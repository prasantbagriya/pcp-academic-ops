import type { Metadata } from "next";
import { LegalDocumentLayout, type LegalSection } from "@/components/LegalDocumentLayout";

export const metadata: Metadata = {
  title: "Privacy Policy — PCP Academic Ops",
  description:
    "Privacy Policy for PCP Academic Ops (scheduler.coachingsinsikar.com & scheduler.app), operated by Prince Eduhub, Sikar.",
};

const PRIVACY_SECTIONS: LegalSection[] = [
  {
    id: "scope",
    title: "Scope & Data Controller",
    paragraphs: [
      "This Privacy Policy explains how Prince Eduhub (PCP Academic Ops), Sikar, Rajasthan collects, processes, stores, and protects operational and account information across the web portal (https://scheduler.coachingsinsikar.com) and associated mobile applications using bundle/package identifier scheduler.app.",
      "This platform is an internal institutional workforce and academic scheduling system strictly for authorized faculty members, floor incharges, building managers, schedulers, and academic administrators.",
    ],
  },
  {
    id: "data-collected",
    title: "Information We Collect",
    paragraphs: [
      "We collect only the information required to operate timetable scheduling, classroom attendance monitoring, duty-hour accounting, and account security:",
    ],
    bullets: [
      "Identity & Directory Profile: Full name, institutional email address, registered mobile phone number, employee/faculty code, campus/wing, building/floor assignment, subject specialization, and an optional compressed profile photograph (client-compressed below 20 KB).",
      "Academic Operations & Attendance Records: OCS timetable assignments, Faculty DPR task logs, Floor Manager classroom entry/exit timestamps, arrangement/substitute records, Teacher End-of-Day (EOD) completion summaries, and resolution/objection submissions.",
      "Device Push Registration Tokens: Firebase Cloud Messaging (FCM) device tokens (Web, Android, or iOS) when a signed-in member grants notification permission to receive schedule updates, emergency morning adjustments, or duty alerts.",
      "Technical Diagnostics: Optional error details (page URL, browser/device user agent, viewport dimensions, and optional screenshots) when a member submits a bug report or enquiry through the in-app Support widget.",
      "Usage Analytics Telemetry: Aggregated page/app interaction and performance telemetry via Google Firebase Analytics (Measurement ID: G-KX0D1SQ9KD), strictly for reliability and operational improvements.",
    ],
  },
  {
    id: "how-used",
    title: "How We Use Information",
    paragraphs: [
      "Information is processed exclusively for institutional academic administration:",
    ],
    bullets: [
      "Publishing daily and next-day class schedules across campuses and preventing room, faculty, and batch time overlaps.",
      "Recording verified classroom entry/exit logs, break/lunch window compliance, and teaching duty hours.",
      "Routing Teacher EOD reports, punctuality objections, and escalations to designated Floor Incharges, Building Incharges, and Academic Heads.",
      "Authenticating accounts, delivering one-time passwords (OTP) for password recovery, and sending real-time schedule or notice alerts.",
    ],
  },
  {
    id: "third-party-services",
    title: "Third-Party Infrastructure & Firebase Services",
    paragraphs: [
      "We do not sell personal data, display third-party advertising, or share faculty records with external data brokers. Advertising SDKs are disabled across our mobile configurations.",
      "To deliver secure authentication and notifications, the platform integrates with:",
    ],
    bullets: [
      "Google Firebase (Project: peh-management): Used strictly for Firebase Cloud Messaging (FCM V1) push delivery across Web, Android, and iOS (scheduler.app), Firebase Phone Authentication SMS OTP verification during password reset, and Google Firebase Analytics for aggregated reliability/usage telemetry (no cross-app ad tracking or personalized ads).",
      "Institutional Domain Email & Brevo Relay: Official domain email mailboxes hosted under coachingsinsikar.com (IMAP/SMTP) handle institutional inbox and outbound notices. Brevo transactional messaging is used strictly for automated OTP verification codes and system notifications where configured.",
    ],
  },
  {
    id: "storage-security",
    title: "Security, Access Isolation & Data Retention",
    paragraphs: [
      "All web and API communication runs over encrypted HTTPS/TLS connections with role-based access control (RBAC) and bearer token authentication.",
      "Teacher schedule, EOD, and resolution data is isolated per faculty account so teachers cannot view another teacher's personal schedule or reports. Floor Incharge and Building Incharge views are scoped to their assigned campus/buildings.",
      "Historical timetable, attendance, and audit records are retained for institutional academic governance. If an administrator deactivates a user account, sign-in access is immediately revoked while historical attendance ledgers remain preserved for audit continuity.",
    ],
  },
  {
    id: "account-deletion",
    title: "Account Deletion & Data Retention Policy",
    paragraphs: [
      "Authorized members may request deletion or deactivation of their login account and push notification tokens at any time using the in-app Profile -> Security & Support section or via the public web page at https://scheduler.coachingsinsikar.com/delete-account.",
      "Upon approval by Super Admin, sign-in credentials, active session tokens, device push subscriptions, and optional profile photos are revoked/removed. Because this platform is an institutional workforce scheduling and attendance ledger, historical timetable slots, DPR records, attendance logs, and audit trails are preserved safely for academic governance and compliance.",
    ],
  },
  {
    id: "your-rights-contact",
    title: "Member Controls & Contact Information",
    paragraphs: [
      "Authorized members can update their bio-data or compressed profile photo from the Profile screen, revoke browser/device push notifications at any time via device settings or logout, request account removal at https://scheduler.coachingsinsikar.com/delete-account, or reach Technical Support at https://scheduler.coachingsinsikar.com/support (admin@coachingsinsikar.com).",
    ],
  },
];

export default function PrivacyPolicyPage() {
  return (
    <LegalDocumentLayout
      activePage="privacy"
      title="Privacy Policy"
      subtitle="How PCP Academic Ops (Prince Eduhub, Sikar) handles account data, classroom scheduling records, Firebase push notifications, analytics telemetry, and mobile authentication across scheduler.coachingsinsikar.com and scheduler.app."
      lastUpdated="December 22, 2026"
      sections={PRIVACY_SECTIONS}
    />
  );
}
