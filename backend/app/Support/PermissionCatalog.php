<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UserRole;

final class PermissionCatalog
{
    /**
     * Authoritative list of granular feature/view permissions configurable by Super Admin.
     *
     * @return list<array{key: string, label: string, category: string, description: string}>
     */
    public static function all(): array
    {
        return [
            [
                'key' => 'ocs_scheduler',
                'label' => 'OCS Timetable Scheduler',
                'category' => 'Planning & Scheduling',
                'description' => 'Manage OCS grids, add/edit room slots, check clashes, and publish daily schedules.',
            ],
            [
                'key' => 'faculty_dpr',
                'label' => 'Faculty DPR Directory',
                'category' => 'Planning & Scheduling',
                'description' => 'Inspect all faculty daily timelines, non-OCS duties, and add/remove manual tasks.',
            ],
            [
                'key' => 'building_incharge',
                'label' => 'Building Incharge Oversight',
                'category' => 'Live Operations',
                'description' => 'Inspect live room queues and accountability reports across all Floor Incharges inside assigned building(s).',
            ],
            [
                'key' => 'floor_manager',
                'label' => 'Floor & House Manager Queue',
                'category' => 'Live Operations',
                'description' => 'Monitor live room occupancy, faculty arrival times, and apply direct attendance logs.',
            ],
            [
                'key' => 'teacher_portal',
                'label' => 'Teacher Schedule & EOD',
                'category' => 'Teacher Workspace',
                'description' => 'Access personal daily timetable, past schedule history, and submit EOD syllabus logs.',
            ],
            [
                'key' => 'resolutions_self',
                'label' => 'Submit Own Resolutions',
                'category' => 'Resolutions & Corrections',
                'description' => 'Raise weekly Monday-cutoff schedule/attendance correction requests for own classes.',
            ],
            [
                'key' => 'resolutions_approval',
                'label' => 'Approve Teacher Resolutions',
                'category' => 'Resolutions & Corrections',
                'description' => 'Review pending resolution requests in side-drawer and approve/reject updates.',
            ],
            [
                'key' => 'notices_self',
                'label' => 'View Own Notices & PDFs',
                'category' => 'Notices & Complaints',
                'description' => 'View and acknowledge own notices, complaints, and download personal PDF reports.',
            ],
            [
                'key' => 'notices_dispatch',
                'label' => 'Issue Formal Notices & PDFs',
                'category' => 'Notices & Complaints',
                'description' => 'Issue notices/complaints to any faculty member with Push, Brevo email, and PDF report.',
            ],
            [
                'key' => 'reports_self',
                'label' => 'Personal Visual & Table Reports',
                'category' => 'Reports & Analytics',
                'description' => 'Generate personal Daily, Weekly, Monthly, Yearly & Custom tabular + chart reports.',
            ],
            [
                'key' => 'reports_all_faculty',
                'label' => 'All-Staff & Individual Reports',
                'category' => 'Reports & Analytics',
                'description' => 'Build institute-wide Master Reports & Individual Faculty reports, charts, CSV & Master PDF.',
            ],
            [
                'key' => 'audit_alerts',
                'label' => 'Executive Audit, Clashes & Imports',
                'category' => 'Governance',
                'description' => 'View clash breakdown, low-duty defaulters, legacy Excel imports, and push change logs.',
            ],
            [
                'key' => 'profile_directory',
                'label' => 'All Staff & Faculty Directory',
                'category' => 'Administration',
                'description' => 'View and edit staff/faculty profiles across the organization (disabled for teachers).',
            ],
            [
                'key' => 'user_access_management',
                'label' => 'Users & Access Control',
                'category' => 'Administration',
                'description' => 'Add or remove users, assign roles, and configure module access permissions (wing-scoped for Academic Head).',
            ],
            [
                'key' => 'qa_paper_manager',
                'label' => 'Q & A Manager (Question Paper Review & Approval)',
                'category' => 'Question Papers & Q & A',
                'description' => 'Assign question papers, track teacher submissions, review & approve submitted papers to finalize them, return papers for correction, and issue linked notices.',
            ],
            [
                'key' => 'ca_payroll_approval',
                'label' => 'CA / Accounts CL & Payroll Approval',
                'category' => 'Payroll & Accounts',
                'description' => 'Review monthly teacher penalty-to-CL deduction statements, download PDF notices, and approve or return monthly payroll deductions.',
            ],
            [
                'key' => 'mail_inbox',
                'label' => 'Domain Email Inbox',
                'category' => 'Domain Email',
                'description' => 'Access assigned shared business mailboxes and own linked @domain email inbox inside the portal.',
            ],
            [
                'key' => 'mailbox_management',
                'label' => 'Domain Email Account Manager',
                'category' => 'Domain Email',
                'description' => 'Create, suspend, reset passwords, resize storage quotas, manage forwarders, and assign team access for domain mailboxes.',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_column(self::all(), 'key');
    }

    /**
     * @return list<string>
     */
    public static function defaultsForRole(UserRole $role, bool $isSuperAdmin = false): array
    {
        if ($isSuperAdmin || $role === UserRole::ADMIN_HEAD) {
            return self::keys();
        }

        return match ($role) {
            UserRole::ACADEMIC_HEAD => [
                'ocs_scheduler',
                'faculty_dpr',
                'building_incharge',
                'floor_manager',
                'teacher_portal',
                'resolutions_self',
                'resolutions_approval',
                'notices_self',
                'notices_dispatch',
                'reports_self',
                'reports_all_faculty',
                'audit_alerts',
                'profile_directory',
                'user_access_management',
                'qa_paper_manager',
                'mail_inbox',
            ],
            UserRole::SCHEDULER => [
                'ocs_scheduler',
                'faculty_dpr',
                'reports_all_faculty',
                'reports_self',
                'mail_inbox',
            ],
            UserRole::BUILDING_INCHARGE => [
                'building_incharge',
                'floor_manager',
                'reports_self',
                'mail_inbox',
            ],
            UserRole::FLOOR_INCHARGE => [
                'floor_manager',
                'reports_self',
                'mail_inbox',
            ],
            UserRole::TEACHER => [
                'teacher_portal',
                'resolutions_self',
                'notices_self',
                'reports_self',
                'mail_inbox',
            ],
            UserRole::QA_MANAGER => [
                'qa_paper_manager',
                'notices_self',
                'notices_dispatch',
                'reports_all_faculty',
                'reports_self',
                'mail_inbox',
            ],
            UserRole::CA_ACCOUNTS => [
                'ca_payroll_approval',
                'mail_inbox',
            ],
            UserRole::PLATFORM_OWNER => [
                'support_owner_panel',
            ],
        };
    }
}
