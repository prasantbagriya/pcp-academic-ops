import type { Metadata } from "next";
import { LegalDocumentLayout, type LegalSection } from "@/components/LegalDocumentLayout";

export const metadata: Metadata = {
  title: "Terms of Service — PCP Academic Ops",
  description:
    "Terms of Service for using PCP Academic Ops (scheduler.coachingsinsikar.com & scheduler.app), Prince Eduhub, Sikar.",
};

const TERMS_SECTIONS: LegalSection[] = [
  {
    id: "authorized-use",
    title: "Authorized Institutional Access Only",
    paragraphs: [
      "By accessing https://scheduler.coachingsinsikar.com or the PCP Academic Ops mobile client (scheduler.app), you agree to these Terms of Service on behalf of yourself as an authorized member or representative of Prince Eduhub (PCP), Sikar.",
      "Public self-registration is disabled. Accounts are provisioned, role-scoped, and activated solely by an authorized Super Admin. Sharing login credentials, OTP codes, or bearer tokens with any third party is strictly prohibited.",
    ],
  },
  {
    id: "operational-duties",
    title: "Scheduling, Floor Monitoring & EOD Responsibilities",
    paragraphs: [
      "Each role must use its designated tools strictly in accordance with institutional academic rules:",
    ],
    bullets: [
      "Schedulers & Academic Heads: Maintain accurate Offline Class Schedule (OCS) slots, respect time-overlap conflict shields (faculty, room, and batch checks), and publish timely division updates.",
      "Floor Managers (Floor Incharges): Record classroom arrival, arrangement/substitute details, and exit timings accurately within the active monitoring window (default 30 minutes). Late or missed submissions escalate to Building Incharges with mandatory miss reasons and accountability tracking.",
      "Building Incharges: Review building-level floor compliance, missed-slot escalations, and floor manager performance across assigned buildings.",
      "Teachers: Review daily and published next-day schedules, submit accurate End-of-Day (EOD) task status before the configured daily cutoff or grace window after the teacher's last scheduled class (IST), and file factual resolution objections within the active weekly review window.",
    ],
  },
  {
    id: "data-integrity",
    title: "Integrity of Academic & Attendance Records",
    paragraphs: [
      "Members must not falsify arrival/exit timestamps, trigger unauthorized overlap overrides without operational justification, or attempt to bypass role-based access boundaries, edit locks, or cutoff windows.",
      "All schedule edits, emergency overrides, substitute flags, resolution approvals, and audit trails are permanently logged for institutional compliance.",
    ],
  },
  {
    id: "notifications-otp",
    title: "Communications, OTPs & Push Notifications",
    paragraphs: [
      "You consent to receiving operational schedule notices, urgent classroom change alerts, PDF performance/notice summaries, and password-recovery OTP messages via institutional domain email (coachingsinsikar.com), Brevo transactional relay, SMS OTP (Firebase Authentication), and Firebase Cloud Messaging (FCM) / Web Push notifications while your account remains active.",
    ],
  },
  {
    id: "suspension-termination",
    title: "Deactivation & Preservation of Audit Records",
    paragraphs: [
      "Prince Eduhub administrators may suspend or deactivate any account at any time upon role transfer, policy violation, or end of tenure. Deactivation immediately revokes login and notification tokens while preserving historical timetable, EOD, and monitoring records for academic audit integrity.",
    ],
  },
  {
    id: "ip-liability",
    title: "Intellectual Property & Service Availability",
    paragraphs: [
      "All timetable matrices, PDF/Excel reports, software interfaces, and underlying operational datasets are proprietary to Prince Eduhub (PCP), Sikar and may not be redistributed outside the institution without written approval.",
      "While we maintain continuous uptime and automated backups, Prince Eduhub provides the portal on an operational best-effort basis and may conduct scheduled maintenance or policy updates as required.",
    ],
  },
  {
    id: "governing-law",
    title: "Governing Law & Policy Updates",
    paragraphs: [
      "These Terms are governed by the applicable laws of India with jurisdiction at Sikar, Rajasthan. Continued use of the platform following an update constitutes acceptance of the revised Terms. Support enquiries may be raised at https://scheduler.coachingsinsikar.com/support and account deletion requests at https://scheduler.coachingsinsikar.com/delete-account.",
    ],
  },
];

export default function TermsOfServicePage() {
  return (
    <LegalDocumentLayout
      activePage="terms"
      title="Terms of Service"
      subtitle="Institutional terms governing authorized access, timetable scheduling, floor monitoring, attendance accountability, and electronic notifications on scheduler.coachingsinsikar.com and scheduler.app."
      lastUpdated="December 22, 2026"
      sections={TERMS_SECTIONS}
    />
  );
}
