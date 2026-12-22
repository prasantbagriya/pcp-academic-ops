import type { Metadata } from "next";
import { AccountDeletionRequestForm } from "@/components/AccountDeletionRequestForm";
import { LegalDocumentLayout, type LegalSection } from "@/components/LegalDocumentLayout";

export const metadata: Metadata = {
  title: "Account Deletion Request — PCP Academic Ops",
  description:
    "Request account deletion or deactivation for PCP Academic Ops (scheduler.coachingsinsikar.com & scheduler.app), Prince Eduhub, Sikar.",
};

const DELETE_SECTIONS: LegalSection[] = [
  {
    id: "how-to-request",
    title: "How to Request Account Deletion",
    paragraphs: [
      "Authorized members of Prince Eduhub (PCP Academic Ops) can request permanent deactivation and removal of their sign-in credentials either directly inside the app (Profile -> Security & Support -> Account Deletion) or from this public web page.",
      "If you can no longer sign in, email admin@coachingsinsikar.com with subject 'Account Deletion Request — PCP Academic Ops' along with your full name, registered mobile number, and faculty/staff code. Requests are verified and processed within 7 business days.",
    ],
  },
  {
    id: "what-is-deleted",
    title: "What Data Is Revoked or Removed",
    paragraphs: [
      "Once your request is verified and approved by an authorized Super Admin:",
    ],
    bullets: [
      "Login Access & Active Sessions: Your account is deactivated and all active API/Sanctum login tokens are immediately revoked.",
      "Push Notification Tokens: Firebase Cloud Messaging (FCM) and Web Push device subscriptions are disconnected so no further alerts are delivered.",
      "Optional Personal Profile Data: Optional profile photographs and editable personal bio-data fields can be cleared on request.",
    ],
  },
  {
    id: "what-is-retained",
    title: "What Institutional Records Are Retained",
    paragraphs: [
      "Because PCP Academic Ops is an employer-provisioned workforce scheduling and classroom compliance system, certain historical records must remain archived strictly for institutional academic audits and statutory continuity:",
    ],
    bullets: [
      "Published OCS timetable history, classroom assignment logs, and substitute records.",
      "Floor Manager monitoring timestamps, Teacher EOD teaching summaries, official notices, and resolution/audit trails.",
      "Minimal account reference markers so historical academic reports and payroll/leave ledgers remain accurate.",
    ],
  },
];

export default function DeleteAccountPage() {
  return (
    <LegalDocumentLayout
      activePage="delete"
      title="Account Deletion & Data Removal"
      subtitle="Self-service and administrator-assisted account deletion workflow for PCP Academic Ops (scheduler.coachingsinsikar.com & scheduler.app)."
      lastUpdated="December 22, 2026"
      sections={DELETE_SECTIONS}
    >
      <AccountDeletionRequestForm />
    </LegalDocumentLayout>
  );
}
